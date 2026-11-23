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
 * Simulation harness: runs the real decision code of a CAT Quiz in memory.
 *
 * Selection, strand balancing, stopping, estimation, effort rules, the strand
 * check and the change verdicts are the plugin's own classes; only the
 * candidates and their clock are simulated. Nothing is written to the
 * database. Usage:
 *
 *   php mod/mhcat/cli/simulate.php --cmid=12 --grid=10:88:2.5 --n=10 --timelimit=60 --seed=1
 *   php mod/mhcat/cli/simulate.php --cmid=12 --population=42:15 --size=2000 --seed=1
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_meetinghouse_core\cefr_mapper as gse_scale;
use mod_mhcat\cat_engine;
use mod_mhcat\integrity_analyzer;
use mod_mhcat\irt\ability_estimator;
use mod_mhcat\irt\model_3pl;
use mod_mhcat\item_bank;
use mod_mhcat\progress;
use mod_mhcat\strand_profile;

[$options, $unrecognized] = cli_get_params([
    'cmid' => 0, 'grid' => '', 'n' => 10, 'population' => '', 'size' => 0, 'seed' => 1,
    'quotas' => null, 'k' => null, 'start' => null, 'ceiling' => null, 'timelimit' => null,
    'minitems' => null, 'effortscoring' => null, 'timemodel' => 'central', 'perturb' => false,
    'gap' => '', 'rushers' => 0, 'pauses' => 0, 'retake' => null, 'plant' => '', 'csv' => '',
    'responses' => false, 'help' => false,
], ['h' => 'help']);

if ($options['help'] || empty($options['cmid'])) {
    cli_writeln("Simulate CAT sittings on an activity's items with the plugin's own decision code.
Options:
  --cmid=ID            course module of the CAT Quiz (settings and items)
  --grid=LO:HI:STEP    true GSE points, with --n sittings at each
  --population=M:SD    true GSE drawn from a normal, with --size sittings
  --seed=N             random seed (same seed, same output)
  --quotas, --k, --start (GSE), --ceiling, --timelimit (minutes), --minitems, --effortscoring=0|1
  --timemodel=central|slow|fast
  --perturb            true b = seed + N(0, 0.5), true a uniform 0.6 to 1.6
  --gap=R:-1.0         true ability on one strand shifted (logits)
  --rushers=0.3        share of each sitting answered in 1 to 3 s at chance
  --pauses=2           pauses of 7 to 15 minutes in each sitting
  --retake=GAIN        each candidate sits twice, the second time GAIN GSE higher
  --plant=B:S:SHIFT    true b of one bucket and strand cell moved (logits)
  --csv=PATH           one row per sitting, or per response with --responses (never under /tmp)");
    exit(0);
}

$cm = get_coursemodule_from_id('mhcat', (int) $options['cmid'], 0, false, MUST_EXIST);
$mhcat = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);
if ($options['quotas'] !== null) {
    $mhcat->strandquotas = $options['quotas'];
}
if ($options['k'] !== null) {
    $mhcat->randomesque = (int) $options['k'];
}
if ($options['start'] !== null) {
    $mhcat->startingtheta = ((float) $options['start'] - 50.0) / 10.0;
}
if ($options['ceiling'] !== null) {
    $mhcat->reportceiling = $options['ceiling'];
}
if ($options['timelimit'] !== null) {
    $mhcat->timelimit = (int) round((float) $options['timelimit'] * 60);
}
if ($options['minitems'] !== null) {
    $mhcat->minitems = (int) $options['minitems'];
}
if ($options['effortscoring'] !== null) {
    $mhcat->effortscoring = (int) $options['effortscoring'];
}
$quotas = item_bank::quotas_or_empty($mhcat->strandquotas ?? '');
$total = $quotas ? array_sum($quotas) : (int) $mhcat->maxitems;
$ceiling = gse_scale::normalize_ceiling($mhcat->reportceiling ?? null);
$labels = gse_scale::all_labels($ceiling);
$labelindex = array_flip($labels);
$poolmax = item_bank::pool_max_gse($ceiling);
$items = $DB->get_records('mhcat_items', ['catquizid' => $mhcat->id, 'status' => 1]);
if (!$items) {
    cli_error('The activity has no active items.');
}
if ($options['csv'] !== '' && strpos(realpath(dirname($options['csv'])) ?: '', '/tmp') === 0) {
    cli_error('Write the CSV under the bench work directory, not /tmp.');
}

mt_srand((int) $options['seed']);
$rng = fn(int $n): int => mt_rand(0, $n - 1);
$uniform = fn(): float => (mt_rand() + 0.5) / (mt_getrandmax() + 1.0);
$normal = function () use ($uniform): float {
    return sqrt(-2.0 * log($uniform())) * cos(2.0 * M_PI * $uniform());
};

// True item parameters.
$plant = $options['plant'] !== '' ? explode(':', $options['plant']) : null;
$truth = [];
foreach ($items as $id => $it) {
    $a = (float) $it->discrimination;
    $b = (float) $it->difficulty;
    if ($options['perturb']) {
        $b += 0.5 * $normal();
        $a = 0.6 + $uniform();
    }
    if ($plant && (string) $it->bucket === $plant[0] && (string) $it->strand === strtoupper($plant[1])) {
        $b += (float) $plant[2];
    }
    $truth[$id] = ['a' => $a, 'b' => $b, 'c' => (float) $it->guessing];
}

// Time model of design 6.1.
$model = $options['timemodel'];
$speeds = [[21, 45, 18], [29, 60, 17], [42, 80, 16], [58, 105, 15], [75, 135, 14], [84, 165, 13], [90, 190, 12]];
$scale = $model === 'slow' ? 1.2 : ($model === 'fast' ? 0.8 : 1.0);
$reread = $model === 'fast' ? ['R' => 1.3, 'other' => 1.5] : ['R' => 1.5, 'other' => 1.8];
$itemtime = function (float $truegse, object $item, float $personf) use ($speeds, $scale, $reread, $normal): float {
    foreach ($speeds as [$hi, $wpm, $over]) {
        if ($truegse <= $hi) {
            break;
        }
    }
    $isr = (string) $item->strand === 'R';
    $t = $over + 60.0 * (int) $item->wordcount * ($isr ? $reread['R'] : $reread['other']) / $wpm;
    // Centered so each spread has mean one (exp(s^2/2) correction), as the design's mirror assumes.
    $t *= $personf * exp(0.25 * $normal() - 0.03125);
    $t = min($t, $isr ? 180.0 : 90.0);
    return $t * $scale;
};

// Strand ability gap.
$gap = [];
if ($options['gap'] !== '') {
    [$gs, $gv] = explode(':', $options['gap']);
    $gap[strtoupper($gs)] = (float) $gv;
}

// Candidates.
$people = [];
if ($options['population'] !== '') {
    [$m, $sd] = array_map('floatval', explode(':', $options['population']));
    for ($i = 0; $i < (int) $options['size']; $i++) {
        $people[] = max(10.0, min(90.0, $m + $sd * $normal()));
    }
} else {
    [$lo, $hi, $step] = array_map('floatval', explode(':', $options['grid'] ?: '10:88:2.5'));
    for ($g = $lo; $g <= $hi + 1e-9; $g += $step) {
        for ($i = 0; $i < (int) $options['n']; $i++) {
            $people[] = $g;
        }
    }
}

$estimator = new ability_estimator((float) $mhcat->mintheta, (float) $mhcat->maxtheta, 0.0, cat_engine::PRIOR_SD);
$mapper = new \mod_mhcat\cefr_mapper($mhcat);
$timelimit = (int) ($mhcat->timelimit ?? 0);
$k = max(1, (int) ($mhcat->randomesque ?? 5));
$effortscoring = !isset($mhcat->effortscoring) || (int) $mhcat->effortscoring;

// One sitting.
$sit = function (
    float $truegse,
    array $earlier
) use (
    $items,
    $truth,
    $quotas,
    $poolmax,
    $k,
    $timelimit,
    $mhcat,
    $estimator,
    $rng,
    $uniform,
    $normal,
    $itemtime,
    $gap,
    $options,
    $effortscoring,
    $mapper,
    $total
) {
    $theta = (float) $mhcat->startingtheta;
    $se = cat_engine::PRIOR_SD;
    $ll = ability_estimator::empty_loglik();
    $responses = [];
    $plain = [];
    $now = 0;
    $cutoff = false;
    $reason = null;
    $personf = exp(0.2 * $normal() - 0.02);
    $truetheta = ($truegse - 50.0) / 10.0;
    $rushset = [];
    if ($options['rushers'] > 0) {
        foreach (range(1, $total) as $pos) {
            if ($uniform() < (float) $options['rushers']) {
                $rushset[$pos] = true;
            }
        }
    }
    $pauseat = [];
    for ($p = 0; $p < (int) $options['pauses']; $p++) {
        $pauseat[mt_rand(2, max(2, $total - 1))] = 420 + mt_rand(0, 480);
    }
    while (true) {
        $d = cat_engine::decide_next([
            'items' => $items, 'quotas' => $quotas, 'responses' => $responses, 'theta' => $theta, 'se' => $se,
            'earlier' => $earlier, 'poolmaxgse' => $poolmax, 'k' => $k, 'timelimit' => $timelimit,
            'deadline' => $timelimit, 'now' => $now, 'sethreshold' => (float) $mhcat->sethreshold,
            'minitems' => (int) $mhcat->minitems, 'maxitems' => (int) $mhcat->maxitems, 'rng' => $rng,
        ]);
        if ($d['stop']) {
            $reason = $d['reason'];
            break;
        }
        $item = $d['item'];
        $pos = count($responses) + 1;
        $tr = $truth[$item->id];
        // Server times are whole seconds: the difference of two integer clock
        // readings, so an answer of t seconds records as floor(t + u).
        if (isset($rushset[$pos])) {
            $sec = (int) floor(1.0 + 2.0 * $uniform() + $uniform());
            $correct = $uniform() < 0.25 ? 1 : 0;
        } else {
            $sec = (int) floor($itemtime($truegse, $item, $personf) + $uniform());
            $th = $truetheta + ($gap[(string) $item->strand] ?? 0.0);
            $correct = $uniform() < model_3pl::probability($th, $tr['a'], $tr['b'], $tr['c']) ? 1 : 0;
        }
        $sec += $pauseat[$pos] ?? 0;
        $sec = max(1, $sec);
        if ($timelimit && $now + $sec > $timelimit + cat_engine::GRACE) {
            $cutoff = true;
            $now = $timelimit;
            $reason = 'time_expired';
            break;
        }
        $now += $sec;
        ability_estimator::add_response(
            $ll,
            (float) $item->discrimination,
            (float) $item->difficulty,
            (float) $item->guessing,
            $correct
        );
        $est = $estimator->estimate_from_loglik($ll);
        $theta = $est['theta'];
        $se = $est['se'];
        $responses[] = (object) ['itemid' => (int) $item->id, 'questionid' => (int) $item->questionid,
            'strand' => (string) $item->strand, 'passagekey' => $item->passagekey, 'seconds' => $sec];
        $plain[] = (object) ['a' => (float) $item->discrimination, 'b' => (float) $item->difficulty,
            'c' => (float) $item->guessing, 'correct' => $correct, 'seconds' => $sec,
            'wordcount' => (int) $item->wordcount, 'strand' => (string) $item->strand,
            'itemid' => (int) $item->id, 'rushed' => isset($rushset[$pos])];
        if ($timelimit && $now >= $timelimit) {
            $reason = 'time_expired';
            break;
        }
    }
    $answered = count($plain);
    if ($answered === 0) {
        return ['answered' => 0, 'reason' => $reason, 'minutes' => 2.0, 'cutoff' => $cutoff];
    }
    $score = cat_engine::final_score($plain, $effortscoring, $estimator);
    foreach ($plain as $i => $r) {
        $r->scored = $score['scored'][$i];
    }
    $effort = integrity_analyzer::effort_flags($plain, ['answered' => $answered, 'total' => $total,
        'minitems' => (int) $mhcat->minitems, 'stopreason' => $reason, 'duration' => $now,
        'effortscoring' => $effortscoring]);
    $placement = $mapper->get_placement($score['theta'], $score['se']);
    $strands = strand_profile::compute(
        $plain,
        $score['theta'],
        (float) $mhcat->mintheta,
        (float) $mhcat->maxtheta,
        array_keys($quotas),
        strand_profile::bound($score['theta'], (float) $mhcat->mintheta, (float) $mhcat->maxtheta, $placement)
    );
    $counts = [];
    $passages = [];
    $violations = 0;
    foreach ($responses as $r) {
        $counts[$r->strand] = ($counts[$r->strand] ?? 0) + 1;
        if (!empty($r->passagekey)) {
            if (isset($passages[$r->passagekey])) {
                $violations++;
            }
            $passages[$r->passagekey] = true;
        }
    }
    foreach ($quotas as $code => $q) {
        $counts[$code] = $counts[$code] ?? 0;
    }
    return [
        'answered' => $answered, 'reason' => $reason, 'minutes' => $now / 60.0 + 2.0, 'cutoff' => $cutoff,
        'theta' => $score['theta'], 'se' => $score['se'], 'placement' => $placement, 'effort' => $effort,
        'strands' => $strands, 'counts' => $counts, 'violations' => $violations,
        'items' => array_column($responses, 'itemid'), 'questions' => array_column($responses, 'questionid'),
        'plain' => $plain,
    ];
};

$qnames = [];
if ($options['responses']) {
    [$qin, $qparams] = $DB->get_in_or_equal(array_values(array_map(fn($it) => (int) $it->questionid, $items)));
    $qnames = $DB->get_records_select_menu('question', "id $qin", $qparams, '', 'id, name');
}

// Run.
$results = [];
$exposure = [];
$csvrows = [];
foreach ($people as $pi => $truegse) {
    $r = $sit($truegse, []);
    $r['true'] = $truegse;
    if ($options['retake'] !== null && $r['answered'] > 0) {
        $second = $sit(min(90.0, $truegse + (float) $options['retake']), array_fill_keys($r['questions'], true));
        $r['retake'] = $second;
    }
    foreach ($r['items'] ?? [] as $iid) {
        $exposure[$iid] = ($exposure[$iid] ?? 0) + 1;
    }
    if ($options['csv'] !== '') {
        if ($options['responses']) {
            foreach ($r['plain'] ?? [] as $seq => $p) {
                $it = $items[$p->itemid];
                $csvrows[] = ['sim', $mhcat->id, $pi + 1, 'completed', '', $r['reason'], '', '',
                    round($r['theta'], 4), round($r['se'], 4), $seq + 1, $it->questionid, $qnames[$it->questionid] ?? '',
                    $p->strand, $it->gse, (string) $it->bucket, (string) $it->calibstatus, $p->a, $p->b, $p->c,
                    $p->correct, '', '', '', '', $p->seconds, '', (int) ($r['effort']['rapid'][$seq] ?? 0),
                    $p->scored ?? 1, '', '', '', round($truegse, 2)];
            }
        } else {
            $csvrows[] = [$pi + 1, round($truegse, 2), $r['answered'], $r['reason'], round($r['minutes'], 2),
                isset($r['theta']) ? round(50 + 10 * $r['theta'], 2) : '', isset($r['se']) ? round(10 * $r['se'], 2) : '',
                $r['placement']['cefr_sub'] ?? '', $r['effort'] ? integrity_analyzer::flag_codes($r['effort']['flags']) : ''];
        }
    }
    unset($r['plain']);
    $results[] = $r;
}

// Report.
$pct = function (array $v, float $p): ?float {
    if (!$v) {
        return null;
    }
    sort($v);
    $idx = ($p / 100) * (count($v) - 1);
    $lo = (int) floor($idx);
    $hi = (int) ceil($idx);
    return $v[$lo] + ($v[$hi] - $v[$lo]) * ($idx - $lo);
};
$fmt = fn($x, $d = 1) => $x === null ? '-' : number_format((float) $x, $d);
$truelabel = function (float $g) use ($ceiling) {
    return gse_scale::gse_to_level($g, $ceiling)['label'];
};
$group = function (float $g) use ($ceiling): string {
    $l = gse_scale::gse_to_level($g, $ceiling);
    if ($l['band'] === 'Pre-A1' || $l['label'] === 'B2+' || !empty($l['above'])) {
        return $l['label'];
    }
    if ($l['band'] === 'B2') {
        return 'B2- and B2';
    }
    return $l['band'];
};

$n = count($results);
$err = [];
$bygroup = [];
$cover = 0;
$exact = 0;
$within1 = 0;
$callright = 0;
$callbinary = 0;
$calln = 0;
$bandmins = [];
$imbal = 0;
$viol = 0;
$mins = [];
$all = 0;
$reasons = [];
$cut = 0;
$rapidflag = 0;
$pauseflag = 0;
$flaggedany = 0;
$strandfalse = [];
$strandn = [];
$verdicts = ['gain' => 0, 'drop' => 0, 'within' => 0];
$aboveverdicts = ['gain' => 0, 'drop' => 0, 'within' => 0];
$overlap = 0;
$scored = 0;
foreach ($results as $r) {
    $reasons[$r['reason']] = ($reasons[$r['reason']] ?? 0) + 1;
    $mins[] = $r['minutes'];
    if ($r['cutoff']) {
        $cut++;
    }
    if ($r['answered'] >= $total) {
        $all++;
    }
    if ($r['answered'] === 0) {
        continue;
    }
    $scored++;
    $est = 50.0 + 10.0 * $r['theta'];
    $e = $est - $r['true'];
    $err[] = $e;
    $g = $group($r['true']);
    $bygroup[$g][] = $e;
    if (abs($e) <= 1.96 * 10.0 * $r['se']) {
        $cover++;
    }
    $tl = $truelabel($r['true']);
    $el = $r['placement']['cefr_sub'];
    $dist = abs(($labelindex[$tl] ?? 0) - ($labelindex[$el] ?? 0));
    $exact += $dist === 0 ? 1 : 0;
    $within1 += $dist <= 1 ? 1 : 0;
    if ($r['true'] >= 67 && $r['true'] <= 88) {
        $calln++;
        $callright += ($tl === $el) ? 1 : 0;
        $trueabove = !empty(gse_scale::gse_to_level($r['true'], $ceiling)['above']);
        $callbinary += ($trueabove === (bool) $r['placement']['above']) ? 1 : 0;
    }
    $bandmins[$group($r['true'])][] = $r['minutes'];
    if ($r['counts']) {
        $imbal = max($imbal, max($r['counts']) - min($r['counts']));
    }
    $viol += $r['violations'];
    $types = array_column($r['effort']['flags'], 'type');
    $isr = in_array('rapid_answers', $types, true) || in_array('mostly_rapid', $types, true);
    $rapidflag += $isr ? 1 : 0;
    $pauseflag += in_array('long_pauses', $types, true) ? 1 : 0;
    foreach ($r['strands'] as $code => $row) {
        if ($row['checkflag'] === 'toofew') {
            continue;
        }
        $strandn[$code] = ($strandn[$code] ?? 0) + 1;
        if ($row['checkflag'] !== 'inline') {
            $strandfalse[$code] = ($strandfalse[$code] ?? 0) + 1;
        }
    }
    if (isset($r['retake']) && $r['retake']['answered'] > 0) {
        $s = $r['retake'];
        $overlap += count(array_intersect($r['questions'], $s['questions']));
        $v = progress::verdict($r['placement']['raw_gse'], 10 * $r['se'], $s['placement']['raw_gse'], 10 * $s['se']);
        $verdicts[$v['verdict']]++;
        if ($r['placement']['above'] && $s['placement']['above']) {
            $aboveverdicts[$v['verdict']]++;
        }
    }
}
$rmse = fn(array $v) => $v ? sqrt(array_sum(array_map(fn($x) => $x * $x, $v)) / count($v)) : null;
$mean = fn(array $v) => $v ? array_sum($v) / count($v) : null;

cli_writeln("Sittings: $n (scored $scored), questions per full sitting: $total, pool limit GSE " . ($poolmax ?? 'none')
    . ", k $k, start GSE " . $fmt(50 + 10 * (float) $mhcat->startingtheta) . ', time limit '
    . ($timelimit ? ($timelimit / 60) . ' min' : 'none') . ", time model $model, seed " . (int) $options['seed']);
cli_writeln('Recovery: bias ' . $fmt($mean($err), 2) . ' GSE, RMSE ' . $fmt($rmse($err), 2) . ' GSE, 95% coverage '
    . $fmt(100 * $cover / max(1, $scored)) . '%');
$order = array_merge(
    ['Pre-A1-', 'Pre-A1', 'Pre-A1+', 'A1', 'A2', 'B1', 'B2- and B2', 'B2+'],
    $ceiling ? ['Above ' . $ceiling] : ['C1', 'C2']
);
foreach ($order as $g) {
    if (!empty($bygroup[$g])) {
        cli_writeln(sprintf(
            '  %-12s n %4d  bias %6s  RMSE %5s',
            $g,
            count($bygroup[$g]),
            $fmt($mean($bygroup[$g]), 2),
            $fmt($rmse($bygroup[$g]), 2)
        ));
    }
}
cli_writeln('Sub-level: exact ' . $fmt(100 * $exact / max(1, $scored)) . '%, within one '
    . $fmt(100 * $within1 / max(1, $scored)) . '%');
cli_writeln('Top call (true GSE 67 to 88): above-or-not right ' . ($calln ? $fmt(100 * $callbinary / $calln) . '%' : '-')
    . ', exact label ' . ($calln ? $fmt(100 * $callright / $calln) . "% of $calln" : '-'));
cli_writeln("Strand balance: largest imbalance $imbal; passage violations $viol");
if ($exposure) {
    $rates = array_map(fn($c) => $c / $n, $exposure);
    $inpool = 0;
    foreach ($items as $it) {
        if ($poolmax === null || \mod_mhcat\irt\item_selector::item_gse($it) <= $poolmax + 1e-9) {
            $inpool++;
        }
    }
    cli_writeln('Exposure: largest rate ' . $fmt(max($rates), 2) . ', over 0.30: '
        . count(array_filter($rates, fn($x) => $x > 0.30)) . ', over 0.20: '
        . count(array_filter($rates, fn($x) => $x > 0.20)) . ', unused in pool: ' . ($inpool - count($exposure)));
}
ksort($reasons);
$rs = [];
foreach ($reasons as $key => $c) {
    $rs[] = "$key " . $fmt(100 * $c / $n) . '%';
}
cli_writeln('Time (minutes, with 2 for the start page): P10 ' . $fmt($pct($mins, 10)) . ', P50 ' . $fmt($pct($mins, 50))
    . ', P90 ' . $fmt($pct($mins, 90)) . "; answered all $total: " . $fmt(100 * $all / $n) . '%; cut off on screen: '
    . $fmt(100 * $cut / $n, 2) . '%');
cli_writeln('Stop reasons: ' . implode(', ', $rs));
$bm = [];
foreach ($order as $g) {
    if (!empty($bandmins[$g])) {
        $bm[] = $g . ' ' . $fmt($pct($bandmins[$g], 50));
    }
}
cli_writeln('Median minutes by true level: ' . implode(', ', $bm));
cli_writeln('Effort: flagged rapid ' . $fmt(100 * $rapidflag / max(1, $scored), 2) . '%, flagged pauses '
    . $fmt(100 * $pauseflag / max(1, $scored), 2) . '%');
$sf = [];
foreach ($strandn as $code => $c) {
    $sf[] = "$code " . $fmt(100 * ($strandfalse[$code] ?? 0) / $c, 2) . '%';
}
cli_writeln('Strand check marked (lower or higher): ' . implode(', ', $sf));
if ($options['retake'] !== null) {
    $vt = array_sum($verdicts);
    cli_writeln("Retakes ($vt pairs): shared questions $overlap; gain " . $fmt(100 * $verdicts['gain'] / max(1, $vt))
        . '%, drop ' . $fmt(100 * $verdicts['drop'] / max(1, $vt)) . '%, within ' . $fmt(100 * $verdicts['within'] / max(1, $vt))
        . '%');
    $at = array_sum($aboveverdicts);
    cli_writeln("  both above the ceiling ($at pairs): gain " . $fmt(100 * $aboveverdicts['gain'] / max(1, $at))
        . '%, drop ' . $fmt(100 * $aboveverdicts['drop'] / max(1, $at)) . '%, within '
        . $fmt(100 * $aboveverdicts['within'] / max(1, $at)) . '%');
}
if ($options['csv'] !== '') {
    $fh = fopen($options['csv'], 'w');
    fputcsv($fh, $options['responses']
        ? array_merge(\mod_mhcat\calibration_export::headers(), ['true_gse'])
        : ['sitting', 'true_gse', 'answered', 'stop_reason', 'minutes', 'est_gse', 'se_gse', 'level', 'flags'], ',', '"', '\\');
    foreach ($csvrows as $row) {
        fputcsv($fh, $row, ',', '"', '\\');
    }
    fclose($fh);
    cli_writeln('CSV: ' . $options['csv'] . ' (' . count($csvrows) . ' rows)');
}
