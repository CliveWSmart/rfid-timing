<?php
// Results and CSV export. Included by api.php (after lib.php and $action are set). Read-only.
declare(strict_types=1);
require_once __DIR__ . '/results_lib.php';
require_once __DIR__ . '/tags_lib.php';

if (!in_array($action, ['results', 'results_csv'], true)) {
    return;
}

// Load everything compute_results() needs for one event. Returns the full response structure.
function load_results(PDO $pdo, int $eventId): array {
    $st = $pdo->prepare('SELECT id, name, date, gun_ms, end_ms, pass_gap_ms, min_time_ms, merge_window_ms FROM events WHERE id = ?');
    $st->execute([$eventId]);
    $event = $st->fetch();
    if (!$event) {
        json_out(['ok' => false, 'error' => 'unknown event'], 404);
    }
    $st = $pdo->prepare("SELECT DISTINCT l.reader_id FROM timing_points tp JOIN timing_point_readers l ON l.timing_point_id = tp.id "
                      . "WHERE tp.event_id = ? AND tp.kind = 'finish' ORDER BY l.reader_id");
    $st->execute([$eventId]);
    $finishReaders = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

    $people = [];
    $st = $pdo->prepare('SELECT bib, name, gender, category FROM participants WHERE event_id = ? ORDER BY bib');
    $st->execute([$eventId]);
    foreach ($st as $p) {
        $people[(int)$p['bib']] = ['bib' => (int)$p['bib'], 'name' => $p['name'], 'gender' => $p['gender'], 'category' => $p['category']];
    }

    $out = ['ok' => true, 'now_ms' => now_ms(), 'event' => $event, 'finish_readers' => $finishReaders,
            'status' => 'ok', 'participants' => count($people), 'finished' => [], 'no_result' => [], 'unmatched' => []];
    if (!$finishReaders) {
        $out['status'] = 'no_finish_point';
        return $out;
    }
    if ($event['gun_ms'] === null) {
        $out['status'] = 'not_started';
        return $out;
    }

    $tagMap = array_map(fn($t) => $t['bib'], event_tag_map($pdo, $eventId));
    $marks = implode(',', array_fill(0, count($finishReaders), '?'));
    $sql = "SELECT reader_id, epc, first_ms, last_ms, read_count FROM passes WHERE reader_id IN ($marks) AND first_ms >= ?";
    $args = [...$finishReaders, (int)$event['gun_ms']];
    if ($event['end_ms'] !== null) {
        $sql .= ' AND first_ms <= ?';
        $args[] = (int)$event['end_ms'];
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $passes = array_map(fn($p) => ['reader_id' => (int)$p['reader_id'], 'epc' => $p['epc'], 'first_ms' => (int)$p['first_ms'],
                                   'last_ms' => (int)$p['last_ms'], 'read_count' => (int)$p['read_count']], $st->fetchAll());

    return array_merge($out, compute_results($event, $passes, $tagMap, $people, $finishReaders));
}

try {
    $pdo = db();     // read-only is enough
    $eventId = (int)($_GET['event_id'] ?? 0);

    if ($action === 'results') {
        json_out(load_results($pdo, $eventId));
    }

    // results_csv: finishers, in order, as a download. UTF-8 with a byte order mark so Excel shows accents.
    $r = load_results($pdo, $eventId);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($r['event']['name'])), '-') ?: 'event';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="results-' . $slug . ($r['event']['date'] ? '-' . $r['event']['date'] : '') . '.csv"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
    $fh = fopen('php://output', 'w');
    fputcsv($fh, ['position', 'bib', 'name', 'gender', 'category', 'time', 'finish_clock_time', 'readers_seen', 'extra_crossings'], ',', '"', '');
    foreach ($r['finished'] as $f) {
        // South African time of day (UTC+2, no daylight saving) of the finish crossing
        $local = $f['crossing_ms'] + 2 * 3600000;
        $clock = gmdate('H:i:s', intdiv($local, 1000)) . '.' . sprintf('%03d', $local % 1000);
        fputcsv($fh, [$f['position'], $f['bib'], $f['name'], $f['gender'], $f['category'], $f['time'], $clock,
                      count($f['readers']) . ' of ' . count($r['finish_readers']), $f['extra_crossings']], ',', '"', '');
    }
    fclose($fh);
    exit;
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}
