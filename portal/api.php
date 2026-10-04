<?php
// JSON endpoint used by the page scripts.
//   GET  api.php?a=poll   reader status + reads/sec + latest passes (called every second)
//   POST api.php?a=cmd    {reader_id, op, args} -> forwarded to the collector
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/tags_lib.php';

const RATE_WINDOW_MS = 5000;   // reads/sec is averaged over this window
const PASS_LIMIT = 50;
// Only these collector operations may be requested from the browser.
const OPS = ['power', 'frequency', 'scantime', 'mode', 'beep', 'inventory', 'read-tid'];

$action = $_GET['a'] ?? '';

if ($action === 'poll' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    [$status, $res] = collector('GET', '/readers', null, 3);
    $out = [
        'now_ms' => (int)(microtime(true) * 1000),
        'collector_ok' => $status === 200 && !empty($res['ok']),
        'readers' => $status === 200 ? ($res['readers'] ?? []) : [],
        'clock' => $status === 200 ? ($res['clock'] ?? null) : null,
        'rates' => new stdClass(),
        'passes' => [],
        'event' => null,
        'db_error' => null,
    ];
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT reader_id, COUNT(*) AS n FROM raw_reads WHERE ts_utc_ms > ? GROUP BY reader_id');
        $st->execute([$out['now_ms'] - RATE_WINDOW_MS]);
        $rates = [];
        foreach ($st as $row) {
            $rates[(string)$row['reader_id']] = round($row['n'] / (RATE_WINDOW_MS / 1000), 1);
        }
        $out['rates'] = (object)$rates;
        $names = $pdo->query('SELECT id, name FROM readers')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($out['readers'] as &$rd) {
            $rd['name'] = $names[$rd['id']] ?? $rd['name'];
        }
        unset($rd);
        // Name the people from the current event's tag links. Unlinked tags stay anonymous (EPC only).
        $eventId = current_event_id($pdo);
        $tagMap = $eventId === null ? [] : event_tag_map($pdo, $eventId);
        if ($eventId !== null) {
            $out['event'] = $pdo->query('SELECT id, name FROM events WHERE id = ' . $eventId)->fetch();
        }
        $st = $pdo->query('SELECT reader_id, epc, first_ms, last_ms, read_count FROM passes '
                        . 'ORDER BY last_ms DESC LIMIT ' . PASS_LIMIT);
        foreach ($st as $row) {
            $row['bib'] = $tagMap[$row['epc']]['bib'] ?? null;
            $row['name'] = $tagMap[$row['epc']]['name'] ?? null;
            $out['passes'][] = $row;
        }
    } catch (Throwable $e) {
        $out['db_error'] = $e->getMessage();
    }
    json_out($out);
}

if ($action === 'cmd') {
    $in = post_json();
    if (!isset($in['reader_id'], $in['op']) || !is_int($in['reader_id'])
            || !is_string($in['op']) || !in_array($in['op'], OPS, true)) {
        json_out(['ok' => false, 'error' => 'need reader_id (int) and op (' . implode('|', OPS) . ')'], 400);
    }
    $args = isset($in['args']) && is_array($in['args']) ? $in['args'] : [];
    [$status, $res] = collector('POST', '/readers/' . $in['reader_id'] . '/' . $in['op'], $args);
    if ($status === 0) {
        json_out(['ok' => false, 'error' => 'collector is not running'], 503);
    }
    if ($in['op'] === 'inventory' && !empty($res['ok']) && !empty($res['confirmed']['tags'])) {
        // Test read: show who each tag is linked to (current event), instead of the collector's EPC-as-text guess.
        try {
            $pdo = db();
            $eventId = current_event_id($pdo);
            $tagMap = $eventId === null ? [] : event_tag_map($pdo, $eventId);
        } catch (Throwable $e) {
            $tagMap = [];
        }
        foreach ($res['confirmed']['tags'] as &$tag) {
            $tag['bib'] = $tagMap[$tag['epc']]['bib'] ?? null;
            $tag['name'] = $tagMap[$tag['epc']]['name'] ?? null;
        }
        unset($tag);
    }
    json_out($res ?? ['ok' => false, 'error' => 'bad reply from collector'], $status);
}

// ---- events (Phase 3). All writes are POST + same-origin; times are UTC milliseconds.
require __DIR__ . '/events_api.php';
require __DIR__ . '/participants_api.php';
require __DIR__ . '/results_api.php';
require __DIR__ . '/readers_api.php';

json_out(['ok' => false, 'error' => 'not found'], 404);
