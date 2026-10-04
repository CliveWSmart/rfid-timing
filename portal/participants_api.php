<?php
// Participant and tag-override actions. Included by api.php (after lib.php and $action are set).
declare(strict_types=1);
require_once __DIR__ . '/participants_lib.php';
require_once __DIR__ . '/tags_lib.php';

const PARTICIPANT_ACTIONS = ['participants', 'participants_import', 'participant_add', 'participant_delete', 'tag_read', 'tag_unlink'];
if (!in_array($action, PARTICIPANT_ACTIONS, true)) {
    return;
}

try {
    $pdo = db_rw();

    if ($action === 'participants') {
        $eventId = (int)($_GET['event_id'] ?? 0);
        $st = $pdo->prepare('SELECT id, bib, name, gender, category FROM participants WHERE event_id = ? ORDER BY bib');
        $st->execute([$eventId]);
        $people = $st->fetchAll();
        // Attach each participant's linked tags (EPC, TID and whether it is a permanent tag).
        $tags = $pdo->prepare('SELECT et.bib, et.epc, t.tid, t.kind FROM event_tags et LEFT JOIN tags t ON t.epc = et.epc '
                            . 'WHERE et.event_id = ? ORDER BY et.linked_ms');
        $tags->execute([$eventId]);
        $byBib = [];
        foreach ($tags as $t) {
            $byBib[$t['bib']][] = ['epc' => $t['epc'], 'tid' => $t['tid'], 'kind' => $t['kind'] ?? 'event'];
        }
        foreach ($people as &$person) {
            $person['tags'] = $byBib[$person['bib']] ?? [];
        }
        unset($person);
        json_out(['ok' => true, 'participants' => $people]);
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
        // Tag links follow the bib, so they survive a re-import. Links to bibs no longer in the list are dropped.
        $drop = $pdo->prepare('DELETE FROM event_tags WHERE event_id = ? AND bib NOT IN (SELECT bib FROM participants WHERE event_id = ?)');
        $drop->execute([$eventId, $eventId]);
        $dropped = $drop->rowCount();
        $pdo->commit();
        json_out(['ok' => true, 'imported' => count($parsed['rows']), 'dropped_links' => $dropped]);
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
        $id = int_field($in, 'id', 1, PHP_INT_MAX);
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM event_tags WHERE (event_id, bib) IN (SELECT event_id, bib FROM participants WHERE id = ?)')->execute([$id]);
        $pdo->prepare('DELETE FROM participants WHERE id = ?')->execute([$id]);
        $pdo->commit();
        json_out(['ok' => true]);
    }

    if ($action === 'tag_read') {
        // Read the tag held against a reader and link it to a participant: one call, so the tag that
        // was read is the tag that gets linked. Refuses unless exactly one tag is in the field.
        $eventId = int_field($in, 'event_id', 1, PHP_INT_MAX);
        $bib = int_field($in, 'bib', 1, 999999);
        $readerId = int_field($in, 'reader_id', 1, 1000);
        $permanent = ($in['permanent'] ?? false) === true;
        if ($busy = reader_is_timing($pdo, $readerId)) {
            json_out(['ok' => false, 'error' => "Reader $readerId is timing the running event \"$busy\". Reading a tag would pause timing: "
                                               . 'use a different reader, or end the event first.'], 400);
        }
        [$status, $res] = collector('POST', "/readers/$readerId/inventory", ['tid' => true], 20);
        if ($status === 0) {
            json_out(['ok' => false, 'error' => 'The collector is not running.'], 503);
        }
        if ($status !== 200 || empty($res['ok'])) {
            json_out(['ok' => false, 'error' => 'Reader error: ' . ($res['error'] ?? "HTTP $status")], 502);
        }
        $found = $res['confirmed']['tags'] ?? [];
        if (count($found) === 0) {
            json_out(['ok' => false, 'error' => 'No tag found. Hold the tag closer to the reader and try again.'], 400);
        }
        if (count($found) > 1) {
            json_out(['ok' => false, 'error' => count($found) . ' tags are in the field. Keep only the tag for this participant near the reader.'], 400);
        }
        $epc = strtoupper((string)$found[0]['epc']);
        $tid = isset($found[0]['tid']) && $found[0]['tid'] !== '' ? strtoupper((string)$found[0]['tid']) : null;
        try {
            $r = link_tag($pdo, $eventId, $bib, $epc, $tid, $permanent);
        } catch (LinkException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage(), 'epc' => $epc, 'tid' => $tid], 400);
        }
        json_out(['ok' => true, 'epc' => $epc, 'tid' => $tid, 'already' => $r['already'], 'warnings' => $r['warnings']]);
    }

    if ($action === 'tag_unlink') {
        $epc = strtoupper(preg_replace('/\s+/', '', (string)($in['epc'] ?? '')));
        if (!preg_match('/^[0-9A-F]{2,62}$/', $epc)) {
            json_out(['ok' => false, 'error' => 'epc must be hexadecimal'], 400);
        }
        unlink_tag($pdo, int_field($in, 'event_id', 1, PHP_INT_MAX), $epc);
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
