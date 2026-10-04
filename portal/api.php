<?php
// JSON endpoint used by app.js.
//   GET  api.php?a=poll   reader status + reads/sec + latest passes (called every second)
//   POST api.php?a=cmd    {reader_id, op, args} -> forwarded to the collector
declare(strict_types=1);
require __DIR__ . '/lib.php';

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
        $st = $pdo->query('SELECT reader_id, epc, first_ms, last_ms, read_count FROM passes '
                        . 'ORDER BY last_ms DESC LIMIT ' . PASS_LIMIT);
        foreach ($st as $row) {
            $row['bib'] = epc_to_bib($row['epc']);
            $out['passes'][] = $row;
        }
    } catch (Throwable $e) {
        $out['db_error'] = $e->getMessage();
    }
    json_out($out);
}

if ($action === 'cmd' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Same-origin only: a page on another site must not be able to change reader settings.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $o = parse_url($origin);
        $originHost = ($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '');
        if ($originHost !== ($_SERVER['HTTP_HOST'] ?? '')) {
            json_out(['ok' => false, 'error' => 'cross-origin request refused'], 403);
        }
    }
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in) || !isset($in['reader_id'], $in['op']) || !is_int($in['reader_id'])
            || !is_string($in['op']) || !in_array($in['op'], OPS, true)) {
        json_out(['ok' => false, 'error' => 'need reader_id (int) and op (' . implode('|', OPS) . ')'], 400);
    }
    $args = isset($in['args']) && is_array($in['args']) ? $in['args'] : [];
    [$status, $res] = collector('POST', '/readers/' . $in['reader_id'] . '/' . $in['op'], $args);
    if ($status === 0) {
        json_out(['ok' => false, 'error' => 'collector is not running'], 503);
    }
    json_out($res ?? ['ok' => false, 'error' => 'bad reply from collector'], $status);
}

json_out(['ok' => false, 'error' => 'not found'], 404);
