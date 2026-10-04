<?php
// Results: turn the passes at an event's finish readers into one finish time per participant.
// Pure functions (no database, no output) so every rule can be tested: php tests/test_results.php
//
// Rules (agreed with Clive):
//  * Only LINKED tags count. A tag that is not linked to a participant is listed as "unmatched".
//  * The passes from all finish readers (left, right, overhead) for one participant that touch or
//    start within the merge window of each other are ONE crossing. Its time is the EARLIEST first
//    read. A participant with two tags still gets one crossing.
//  * Result = the first crossing at or after gun time + minimum finish time. Crossings before that
//    are "too early" (ignored); later ones are "extra crossings" (listed, not counted).
//  * Passes that start before the gun time, or after the event's end time, are ignored.
//  * Order by elapsed time; equal times (to the millisecond) share a position.
declare(strict_types=1);

// Elapsed milliseconds as h:mm:ss.t. Tenths are TRUNCATED, never rounded (road-race convention).
function format_elapsed(int $ms): string {
    $ms = max(0, $ms);
    $s = intdiv($ms, 1000);
    return sprintf('%d:%02d:%02d.%d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60, intdiv($ms, 100) % 10);
}

// Group passes (any order) into crossings. A pass joins the current crossing when it starts no later
// than $windowMs after the crossing's latest read, so overlapping passes always join.
function cluster_crossings(array $passes, int $windowMs): array {
    usort($passes, fn($a, $b) => $a['first_ms'] <=> $b['first_ms']);
    $crossings = [];
    foreach ($passes as $p) {
        $n = count($crossings);
        if ($n && $p['first_ms'] <= $crossings[$n - 1]['last_ms'] + $windowMs) {
            $c = &$crossings[$n - 1];
            $c['last_ms'] = max($c['last_ms'], $p['last_ms']);
            $c['passes'][] = $p;
            unset($c);
        } else {
            $crossings[] = ['first_ms' => $p['first_ms'], 'last_ms' => $p['last_ms'], 'passes' => [$p]];
        }
    }
    foreach ($crossings as &$c) {
        $c['readers'] = array_values(array_unique(array_column($c['passes'], 'reader_id')));
        sort($c['readers']);
    }
    return $crossings;
}

// $event: gun_ms, end_ms (nullable), min_time_ms, merge_window_ms
// $passes: [reader_id, epc, first_ms, last_ms, read_count] from the passes table
// $tagMap: epc => bib (tags linked in this event)   $participants: bib => [bib, name, gender, category]
// $finishReaders: reader ids at the event's finish timing points
function compute_results(array $event, array $passes, array $tagMap, array $participants, array $finishReaders): array {
    $gun = (int)$event['gun_ms'];
    $end = $event['end_ms'] === null ? null : (int)$event['end_ms'];
    $minMs = (int)$event['min_time_ms'];
    $window = (int)$event['merge_window_ms'];

    $byBib = [];       // bib => passes
    $unmatched = [];   // epc => passes
    foreach ($passes as $p) {
        if (!in_array((int)$p['reader_id'], $finishReaders, true) || $p['first_ms'] < $gun || ($end !== null && $p['first_ms'] > $end)) {
            continue;
        }
        $bib = $tagMap[$p['epc']] ?? null;
        if ($bib !== null && isset($participants[$bib])) {
            $byBib[$bib][] = $p;
        } else {
            $unmatched[$p['epc']][] = $p;
        }
    }

    $hasTag = [];
    foreach ($tagMap as $bib) {
        $hasTag[$bib] = true;
    }

    $finished = [];
    $noResult = [];
    foreach ($participants as $bib => $person) {
        $crossings = cluster_crossings($byBib[$bib] ?? [], $window);
        $tooEarly = 0;
        $counted = null;
        $extra = 0;
        foreach ($crossings as $c) {
            if ($counted === null) {
                if ($c['first_ms'] - $gun < $minMs) {
                    $tooEarly++;
                } else {
                    $counted = $c;
                }
            } else {
                $extra++;
            }
        }
        if ($counted === null) {
            $reason = !isset($hasTag[$bib]) ? 'no tag linked' : ($tooEarly ? 'only seen before the minimum finish time' : 'not seen at the finish');
            $noResult[] = $person + ['reason' => $reason, 'too_early' => $tooEarly];
            continue;
        }
        $elapsed = $counted['first_ms'] - $gun;
        $finished[] = $person + [
            'crossing_ms' => $counted['first_ms'], 'elapsed_ms' => $elapsed, 'time' => format_elapsed($elapsed),
            'readers' => $counted['readers'], 'reads' => array_sum(array_column($counted['passes'], 'read_count')),
            'extra_crossings' => $extra, 'too_early' => $tooEarly,
        ];
    }

    usort($finished, fn($a, $b) => [$a['elapsed_ms'], $a['bib']] <=> [$b['elapsed_ms'], $b['bib']]);
    $pos = 0;
    $prev = null;
    foreach ($finished as $i => &$f) {
        if ($f['elapsed_ms'] !== $prev) {
            $pos = $i + 1;
            $prev = $f['elapsed_ms'];
        }
        $f['position'] = $pos;
    }
    unset($f);
    usort($noResult, fn($a, $b) => $a['bib'] <=> $b['bib']);

    $unmatchedList = [];
    foreach ($unmatched as $epc => $ps) {
        $unmatchedList[] = [
            'epc' => $epc, 'passes' => count($ps), 'reads' => array_sum(array_column($ps, 'read_count')),
            'first_ms' => min(array_column($ps, 'first_ms')), 'last_ms' => max(array_column($ps, 'last_ms')),
            'readers' => array_values(array_unique(array_column($ps, 'reader_id'))),
        ];
    }
    usort($unmatchedList, fn($a, $b) => $a['first_ms'] <=> $b['first_ms']);

    return ['finished' => $finished, 'no_result' => $noResult, 'unmatched' => $unmatchedList];
}
