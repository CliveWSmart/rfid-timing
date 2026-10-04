<?php
// Participant and tag-override actions. Included by api.php (after lib.php and $action are set).
declare(strict_types=1);
require_once __DIR__ . '/participants_lib.php';

const PARTICIPANT_ACTIONS = ['participants', 'participants_import', 'participant_add', 'participant_delete', 'tag_add', 'tag_delete'];
if (!in_array($action, PARTICIPANT_ACTIONS, true)) {
    return;
}

function hex_field(array $in, string $key, int $minBytes, int $maxBytes, bool $optional = false): ?string {
    $v = $in[$key] ?? null;
    if (($v === null || $v === '') && $optional) {
        return null;
    }
    $v = is_string($v) ? strtoupper(preg_replace('/\s+/', '', $v)) : '';
    if (!preg_match('/^[0-9A-F]+$/', $v) || strlen($v) % 2 || strlen($v) < $minBytes * 2 || strlen($v) > $maxBytes * 2) {
        json_out(['ok' => false, 'error' => "$key must be hexadecimal, $minBytes to $maxBytes bytes (for example 3030303032000000)"], 400);
    }
    return $v;
}

try {
    $pdo = db_rw();

    if ($action === 'participants') {
        $eventId = (int)($_GET['event_id'] ?? 0);
        $st = $pdo->prepare('SELECT id, bib, name, gender, category FROM participants WHERE event_id = ? ORDER BY bib');
        $st->execute([$eventId]);
        $tags = $pdo->query('SELECT epc, tid, bib FROM tag_map ORDER BY bib, epc')->fetchAll();
        json_out(['ok' => true, 'participants' => $st->fetchAll(), 'tags' => $tags]);
    }

    $in = post_json();

    if ($action === 'participants_import') {
        $eventId = int_field($in, 'event_id', 1, PHP_INT_MAX);
        $csv = $in['csv'] ?? null;
        if (!is_string($csv)) {
            json_out(['ok' => false, 'error' => 'csv text is required'], 400);
        }
        $known = $pdo->prepare('SELECT COUNT(*) FROM events WHERE id = ?');
        $known->execute([$eventId]);
        if (!(int)$known->fetchColumn()) {
            json_out(['ok' => false, 'error' => 'unknown event'], 400);
        }
        $parsed = parse_participants_csv($csv);
        if ($parsed['errors']) {
            // Nothing is imported when anything is wrong. Show the first 25 problems.
            json_out(['ok' => false, 'error' => 'The file was not imported.', 'details' => array_slice($parsed['errors'], 0, 25),
                      'more' => max(0, count($parsed['errors']) - 25)], 400);
        }
        // Replaces the event's whole list, atomically: a corrected file can simply be imported again.
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM participants WHERE event_id = ?')->execute([$eventId]);
        $ins = $pdo->prepare('INSERT INTO participants(event_id, bib, name, gender, category) VALUES(?,?,?,?,?)');
        foreach ($parsed['rows'] as $r) {
            $ins->execute([$eventId, $r['bib'], $r['name'], $r['gender'], $r['category']]);
        }
        $pdo->commit();
        json_out(['ok' => true, 'imported' => count($parsed['rows'])]);
    }

    if ($action === 'participant_add') {
        $eventId = int_field($in, 'event_id', 1, PHP_INT_MAX);
        [$r, $errors] = check_participant((string)($in['bib'] ?? ''), (string)($in['name'] ?? ''),
                                          (string)($in['gender'] ?? ''), (string)($in['category'] ?? ''));
        if ($r === null) {
            json_out(['ok' => false, 'error' => $errors[0]], 400);
        }
        $dup = $pdo->prepare('SELECT COUNT(*) FROM participants WHERE event_id = ? AND bib = ?');
        $dup->execute([$eventId, $r['bib']]);
        if ((int)$dup->fetchColumn()) {
            json_out(['ok' => false, 'error' => "bib {$r['bib']} is already in this event"], 400);
        }
        $pdo->prepare('INSERT INTO participants(event_id, bib, name, gender, category) VALUES(?,?,?,?,?)')
            ->execute([$eventId, $r['bib'], $r['name'], $r['gender'], $r['category']]);
        json_out(['ok' => true]);
    }

    if ($action === 'participant_delete') {
        $pdo->prepare('DELETE FROM participants WHERE id = ?')->execute([int_field($in, 'id', 1, PHP_INT_MAX)]);
        json_out(['ok' => true]);
    }

    if ($action === 'tag_add') {
        $epc = hex_field($in, 'epc', 1, 31);
        $tid = hex_field($in, 'tid', 1, 31, true);
        $bib = int_field($in, 'bib', 1, 999999);
        // INSERT OR REPLACE: setting a tag again just changes its bib.
        $pdo->prepare('INSERT OR REPLACE INTO tag_map(epc, tid, bib) VALUES(?,?,?)')->execute([$epc, $tid, $bib]);
        json_out(['ok' => true]);
    }

    if ($action === 'tag_delete') {
        $pdo->prepare('DELETE FROM tag_map WHERE epc = ?')->execute([hex_field($in, 'epc', 1, 31)]);
        json_out(['ok' => true]);
    }
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 503);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['ok' => false, 'error' => 'database error: ' . $e->getMessage()], 500);
}
