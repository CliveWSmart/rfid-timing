<?php
// Tests for the results rules. Run: php tests/test_results.php
declare(strict_types=1);
require __DIR__ . '/../portal/results_lib.php';

$failures = 0;
function check(string $label, $actual, $expected): void {
    global $failures;
    $ok = $actual === $expected;
    echo ($ok ? 'PASS ' : 'FAIL '), $label, "\n";
    if (!$ok) {
        $failures++;
        echo '   expected: ', json_encode($expected), "\n   actual:   ", json_encode($actual), "\n";
    }
}

const GUN = 1_000_000_000_000;          // an arbitrary gun time (UTC ms)
function pass(int $reader, string $epc, int $firstAfterGun, int $spanMs = 500, int $reads = 5): array {
    return ['reader_id' => $reader, 'epc' => $epc, 'first_ms' => GUN + $firstAfterGun,
            'last_ms' => GUN + $firstAfterGun + $spanMs, 'read_count' => $reads];
}
$event = ['gun_ms' => GUN, 'end_ms' => null, 'min_time_ms' => 60000, 'merge_window_ms' => 5000];
$people = [
    1 => ['bib' => 1, 'name' => 'Anna', 'gender' => 'F', 'category' => 'Senior'],
    2 => ['bib' => 2, 'name' => 'Ben', 'gender' => 'M', 'category' => 'Senior'],
    3 => ['bib' => 3, 'name' => 'Cara', 'gender' => 'F', 'category' => 'Junior'],
    4 => ['bib' => 4, 'name' => 'Dan', 'gender' => 'M', 'category' => 'Master'],
];
$tags = ['E1' => 1, 'E2' => 2, 'E3' => 3];   // bib 4 has no tag linked
$finish = [1, 2, 3];
$minute = 60000;

function run(array $event, array $passes, array $tags, array $people, array $finish): array {
    return compute_results($event, $passes, $tags, $people, $finish);
}

// ---- format_elapsed
check('format 0', format_elapsed(0), '0:00:00.0');
check('format truncates, never rounds (59.99 s)', format_elapsed(59999), '0:00:59.9');
check('format 20:34.567', format_elapsed(20 * 60000 + 34567), '0:20:34.5');
check('format over an hour', format_elapsed(3600000 + 2 * 60000 + 3000 + 40), '1:02:03.0');

// ---- the 3-reader example from the design discussion
$r = run($event, [
    pass(1, 'E1', 20 * $minute + 410, 570, 9),     // left
    pass(2, 'E1', 20 * $minute + 350, 750, 12),    // right: earliest
    pass(3, 'E1', 20 * $minute + 520, 180, 4),     // overhead
], $tags, $people, $finish);
check('three readers, one crossing', count($r['finished']), 1);
check('time = earliest first read', $r['finished'][0]['elapsed_ms'], 20 * $minute + 350);
check('time text', $r['finished'][0]['time'], '0:20:00.3');
check('all three readers recorded', $r['finished'][0]['readers'], [1, 2, 3]);
check('reads summed', $r['finished'][0]['reads'], 25);
check('no extras', $r['finished'][0]['extra_crossings'], 0);

// ---- merge window: a gap up to 5 s joins, more than 5 s is a new crossing
$r = run($event, [pass(1, 'E1', 20 * $minute, 1000), pass(2, 'E1', 20 * $minute + 1000 + 5000)], $tags, $people, $finish);
check('start exactly window after the last read joins', [count($r['finished']), $r['finished'][0]['extra_crossings']], [1, 0]);
$r = run($event, [pass(1, 'E1', 20 * $minute, 1000), pass(2, 'E1', 20 * $minute + 1000 + 5001)], $tags, $people, $finish);
check('1 ms later is a second crossing, which is extra', [count($r['finished']), $r['finished'][0]['extra_crossings']], [1, 1]);
check('...and the first crossing still counts', $r['finished'][0]['elapsed_ms'], 20 * $minute);
$r = run($event, [pass(1, 'E1', 20 * $minute, 9000), pass(2, 'E1', 20 * $minute + 8000)], $tags, $people, $finish);
check('a slow runner: overlapping passes join however long', $r['finished'][0]['extra_crossings'], 0);

// ---- minimum finish time
$r = run($event, [pass(1, 'E1', 30000), pass(1, 'E1', 20 * $minute)], $tags, $people, $finish);
check('crossing before the minimum time is ignored, the later one counts', [$r['finished'][0]['elapsed_ms'], $r['finished'][0]['too_early']], [20 * $minute, 1]);
$r = run($event, [pass(1, 'E1', $minute)], $tags, $people, $finish);
check('exactly the minimum time counts', count($r['finished']), 1);
$r = run($event, [pass(1, 'E1', $minute - 1)], $tags, $people, $finish);
check('1 ms under the minimum does not', [count($r['finished']), $r['no_result'][0]['reason']], [0, 'only seen before the minimum finish time']);

// ---- second lap / extra crossings
$r = run($event, [pass(1, 'E1', 20 * $minute), pass(1, 'E1', 41 * $minute)], $tags, $people, $finish);
check('later crossing is extra, first counts', [$r['finished'][0]['elapsed_ms'], $r['finished'][0]['extra_crossings']], [20 * $minute, 1]);

// ---- two tags for one participant
$tags2 = $tags + ['E1b' => 1];
$r = run($event, [pass(1, 'E1', 20 * $minute + 200), pass(2, 'E1b', 20 * $minute)], $tags2, $people, $finish);
check('two tags, one participant, one crossing, earliest wins', [count($r['finished']), $r['finished'][0]['elapsed_ms']], [1, 20 * $minute]);

// ---- ordering and positions
$r = run($event, [
    pass(1, 'E2', 25 * $minute), pass(1, 'E1', 20 * $minute), pass(1, 'E3', 25 * $minute),
], $tags, $people, $finish);
check('ordered by time', array_column($r['finished'], 'bib'), [1, 2, 3]);
check('equal times share a position, next is skipped', array_column($r['finished'], 'position'), [1, 2, 2]);

// ---- who has no result, and why
$r = run($event, [pass(1, 'E1', 20 * $minute)], $tags, $people, $finish);
check('no-result list in bib order', array_column($r['no_result'], 'bib'), [2, 3, 4]);
check('reasons', array_column($r['no_result'], 'reason'), ['not seen at the finish', 'not seen at the finish', 'no tag linked']);

// ---- unlinked tags
$r = run($event, [pass(1, 'EX', 22 * $minute, 500, 7), pass(2, 'EX', 22 * $minute + 100, 500, 3), pass(1, 'E1', 20 * $minute)], $tags, $people, $finish);
check('unlinked tag listed, not counted', [count($r['finished']), count($r['unmatched'])], [1, 1]);
check('unmatched details', [$r['unmatched'][0]['epc'], $r['unmatched'][0]['passes'], $r['unmatched'][0]['reads'], $r['unmatched'][0]['readers']], ['EX', 2, 10, [1, 2]]);
$r = run($event, [pass(1, 'E9', 20 * $minute)], ['E9' => 77] + $tags, $people, $finish);
check('a link to a bib that is not in the list is unmatched', [count($r['finished']), $r['unmatched'][0]['epc']], [0, 'E9']);

// ---- which passes belong to the event
$r = run($event, [pass(1, 'E1', -5000), pass(1, 'E1', 20 * $minute)], $tags, $people, $finish);
check('a pass that started before the gun is ignored', [$r['finished'][0]['elapsed_ms'], $r['finished'][0]['too_early']], [20 * $minute, 0]);
$r = run($event, [pass(3, 'E1', 20 * $minute)], $tags, $people, [1, 2]);
check('a pass at a non-finish reader is ignored', count($r['finished']), 0);
$ended = ['end_ms' => GUN + 90 * $minute] + $event;
$r = run($ended, [pass(1, 'E1', 20 * $minute), pass(1, 'E2', 90 * $minute + 1), pass(1, 'E3', 90 * $minute)], $tags, $people, $finish);
check('passes after the end time are ignored (end itself counts)', array_column($r['finished'], 'bib'), [1, 3]);
check('they do not even appear as unmatched', count($r['unmatched']), 0);

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
