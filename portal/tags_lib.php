<?php
// Linking tags (by EPC) to participants (by bib) for one event. Database logic only, so it can be
// tested from the command line (tests/test_portal.php).
//
// The readers report only the EPC during a race, so the EPC is what identifies a tag. The TID (the
// chip's own serial number, always unique) is stored next to it to catch two tags sharing one EPC.
declare(strict_types=1);

// A problem the user can fix (shown as-is in the portal).
class LinkException extends RuntimeException {}

// Link tag $epc to the participant with bib $bib in event $eventId.
// $permanent = a tag the participant owns (kept in the registry for future events).
// Returns ['already' => bool, 'warnings' => string[]]. Throws LinkException when it must not be linked.
function link_tag(PDO $pdo, int $eventId, int $bib, string $epc, ?string $tid, bool $permanent): array {
    $p = $pdo->prepare('SELECT name FROM participants WHERE event_id = ? AND bib = ?');
    $p->execute([$eventId, $bib]);
    $name = $p->fetchColumn();
    if ($name === false) {
        throw new LinkException("There is no participant with bib $bib in this event.");
    }
    $warnings = [];

    // Two different chips sharing one EPC is the worst case, so it is checked first.
    $reg = $pdo->prepare('SELECT tid, kind, owner FROM tags WHERE epc = ?');
    $reg->execute([$epc]);
    $known = $reg->fetch();
    if ($known && $tid !== null && $known['tid'] !== null && strcasecmp($known['tid'], $tid) !== 0) {
        throw new LinkException('A different tag with the same EPC was registered before (its TID is ' . $known['tid']
                              . ', this one is ' . $tid . '). Two tags sharing an EPC cannot be told apart by the readers: '
                              . 'do not use either of them.');
    }
    if ($known && $known['kind'] === 'permanent' && $known['owner'] !== null && $known['owner'] !== $name) {
        $warnings[] = "This is registered as a permanent tag for {$known['owner']}.";
    }
    // One tag, one participant per event.
    $st = $pdo->prepare('SELECT et.bib, p.name FROM event_tags et LEFT JOIN participants p '
                      . 'ON p.event_id = et.event_id AND p.bib = et.bib WHERE et.event_id = ? AND et.epc = ?');
    $st->execute([$eventId, $epc]);
    $existing = $st->fetch();
    if ($existing && (int)$existing['bib'] === $bib) {
        return ['already' => true, 'warnings' => []];
    }
    if ($existing) {
        throw new LinkException("This tag is already linked to bib {$existing['bib']} ({$existing['name']}) in this event. "
                              . 'Unlink it there first.');
    }

    if ($tid === null) {
        $warnings[] = 'The tag\'s TID could not be read, so duplicate EPCs cannot be checked for this tag.';
    }

    $pdo->beginTransaction();
    try {
        $kind = $permanent ? 'permanent' : 'event';
        $pdo->prepare('INSERT INTO tags(epc, tid, kind, owner, created_ms) VALUES(?,?,?,?,?) '
                    . 'ON CONFLICT(epc) DO UPDATE SET tid = COALESCE(tags.tid, excluded.tid), '
                    . "kind = CASE WHEN excluded.kind = 'permanent' THEN 'permanent' ELSE tags.kind END, "
                    . "owner = CASE WHEN excluded.kind = 'permanent' THEN excluded.owner ELSE tags.owner END")
            ->execute([$epc, $tid, $kind, $permanent ? $name : null, now_ms()]);
        $pdo->prepare('INSERT INTO event_tags(event_id, epc, bib, linked_ms) VALUES(?,?,?,?)')
            ->execute([$eventId, $epc, $bib, now_ms()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['already' => false, 'warnings' => $warnings];
}

function unlink_tag(PDO $pdo, int $eventId, string $epc): void {
    $pdo->prepare('DELETE FROM event_tags WHERE event_id = ? AND epc = ?')->execute([$eventId, $epc]);
}

// epc => ['bib' => int, 'name' => string] for every tag linked in the event.
function event_tag_map(PDO $pdo, int $eventId): array {
    $st = $pdo->prepare('SELECT et.epc, et.bib, p.name FROM event_tags et LEFT JOIN participants p '
                      . 'ON p.event_id = et.event_id AND p.bib = et.bib WHERE et.event_id = ?');
    $st->execute([$eventId]);
    $map = [];
    foreach ($st as $r) {
        $map[$r['epc']] = ['bib' => (int)$r['bib'], 'name' => (string)$r['name']];
    }
    return $map;
}

// The event the Live page and Test read should name people for: the most recently created event that
// is running (gun time set, not ended), otherwise simply the most recent event. null if there are none.
function current_event_id(PDO $pdo): ?int {
    $id = $pdo->query('SELECT id FROM events WHERE gun_ms IS NOT NULL AND end_ms IS NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($id === false) {
        $id = $pdo->query('SELECT id FROM events ORDER BY id DESC LIMIT 1')->fetchColumn();
    }
    return $id === false ? null : (int)$id;
}

// Is this reader a finish reader of an event that is running right now? Reading a tag on it would
// pause timing, so the portal refuses.
function reader_is_timing(PDO $pdo, int $readerId): ?string {
    $st = $pdo->prepare('SELECT e.name FROM events e JOIN timing_points tp ON tp.event_id = e.id '
                      . 'JOIN timing_point_readers l ON l.timing_point_id = tp.id '
                      . 'WHERE l.reader_id = ? AND e.gun_ms IS NOT NULL AND e.end_ms IS NULL LIMIT 1');
    $st->execute([$readerId]);
    $name = $st->fetchColumn();
    return $name === false ? null : (string)$name;
}

// Replace an event's participant list with $rows (from parse_participants_csv) in one transaction, and
// link the permanent tags the CSV lists. Tags linked with "Read tag" are untouched (links follow the bib,
// so a re-import keeps them); links for bibs that are no longer in the list are dropped.
// A tag in the CSV that is already linked to another bib in this event as an EVENT (hire) tag is refused:
// unlink it first. If it is a permanent tag linked to another bib, the CSV wins and the tag moves.
// Returns ['imported', 'tags_linked', 'tags_moved', 'dropped_links']. Throws LinkException on a conflict.
function import_participants(PDO $pdo, int $eventId, array $rows): array {
    $find = $pdo->prepare('SELECT et.bib, COALESCE(t.kind, \'event\') AS kind FROM event_tags et '
                        . 'LEFT JOIN tags t ON t.epc = et.epc WHERE et.event_id = ? AND et.epc = ?');
    foreach ($rows as $r) {
        foreach ($r['tags'] as $epc) {
            $find->execute([$eventId, $epc]);
            $cur = $find->fetch();
            if ($cur && (int)$cur['bib'] !== $r['bib'] && $cur['kind'] !== 'permanent') {
                throw new LinkException("Tag $epc (bib {$r['bib']} in the file) is already linked to bib {$cur['bib']} as an event tag "
                                      . 'in this event. Unlink it on the Participants page first.');
            }
        }
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM participants WHERE event_id = ?')->execute([$eventId]);
        $ins = $pdo->prepare('INSERT INTO participants(event_id, bib, name, gender, category) VALUES(?,?,?,?,?)');
        $reg = $pdo->prepare("INSERT INTO tags(epc, tid, kind, owner, created_ms) VALUES(?, NULL, 'permanent', ?, ?) "
                           . "ON CONFLICT(epc) DO UPDATE SET kind = 'permanent', owner = excluded.owner");
        $del = $pdo->prepare('DELETE FROM event_tags WHERE event_id = ? AND epc = ?');
        $link = $pdo->prepare('INSERT INTO event_tags(event_id, epc, bib, linked_ms) VALUES(?,?,?,?)');
        $linked = 0;
        $moved = 0;
        foreach ($rows as $r) {
            $ins->execute([$eventId, $r['bib'], $r['name'], $r['gender'], $r['category']]);
            foreach ($r['tags'] as $epc) {
                $find->execute([$eventId, $epc]);
                $cur = $find->fetch();
                if ($cur && (int)$cur['bib'] === $r['bib']) {
                    $reg->execute([$epc, $r['name'], now_ms()]);   // already linked here: just make sure it is marked permanent
                    continue;
                }
                if ($cur) {
                    $moved++;
                    $del->execute([$eventId, $epc]);
                }
                $reg->execute([$epc, $r['name'], now_ms()]);
                $link->execute([$eventId, $epc, $r['bib'], now_ms()]);
                $linked++;
            }
        }
        $drop = $pdo->prepare('DELETE FROM event_tags WHERE event_id = ? AND bib NOT IN (SELECT bib FROM participants WHERE event_id = ?)');
        $drop->execute([$eventId, $eventId]);
        $dropped = $drop->rowCount();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['imported' => count($rows), 'tags_linked' => $linked, 'tags_moved' => $moved, 'dropped_links' => $dropped];
}
