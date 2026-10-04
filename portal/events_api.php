<?php
// Event, timing point and gun time actions. Included by api.php (which has already
// loaded lib.php and read $action). Everything here uses the read-write connection.
declare(strict_types=1);

const EVENT_ACTIONS = ['events', 'event_save', 'event_gun', 'event_end', 'tp_save', 'tp_delete'];
if (!in_array($action, EVENT_ACTIONS, true)) {
    return;
}

// Whole-number field from the request, with limits.
function int_field(array $in, string $key, int $lo, int $hi): int {
    $v = $in[$key] ?? null;
    if (!is_int($v) || $v < $lo || $v > $hi) {
        json_out(['ok' => false, 'error' => "$key must be a whole number $lo..$hi"], 400);
    }
    return $v;
}

function load_events(PDO $pdo): array {
    $events = $pdo->query('SELECT id, name, date, gun_ms, end_ms, pass_gap_ms, min_time_ms, merge_window_ms '
                        . 'FROM events ORDER BY id DESC')->fetchAll();
    $tps = $pdo->query('SELECT id, event_id, name, kind, seq FROM timing_points ORDER BY seq, id')->fetchAll();
    $links = $pdo->query('SELECT timing_point_id, reader_id FROM timing_point_readers ORDER BY reader_id')->fetchAll();
    $readersOf = [];
    foreach ($links as $l) {
        $readersOf[$l['timing_point_id']][] = (int)$l['reader_id'];
    }
    $byEvent = [];
    foreach ($tps as $tp) {
        $tp['reader_ids'] = $readersOf[$tp['id']] ?? [];
        $byEvent[$tp['event_id']][] = $tp;
    }
    foreach ($events as &$e) {
        $e['timing_points'] = $byEvent[$e['id']] ?? [];
    }
    return $events;
}

try {
    $pdo = db_rw();

    if ($action === 'events') {
        $readers = $pdo->query('SELECT id, name FROM readers ORDER BY id')->fetchAll();
        json_out(['ok' => true, 'now_ms' => now_ms(), 'events' => load_events($pdo), 'readers' => $readers]);
    }

    $in = post_json();

    if ($action === 'event_save') {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            json_out(['ok' => false, 'error' => 'name is required (max 100 characters)'], 400);
        }
        $date = $in['date'] ?? null;
        if ($date !== null && $date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) {
            json_out(['ok' => false, 'error' => 'date must be YYYY-MM-DD'], 400);
        }
        $date = $date === '' ? null : $date;
        $gap = int_field($in, 'pass_gap_ms', 100, 60000);
        $minTime = int_field($in, 'min_time_ms', 0, 86400000);
        $merge = int_field($in, 'merge_window_ms', 0, 600000);
        if (isset($in['id'])) {
            $st = $pdo->prepare('UPDATE events SET name=?, date=?, pass_gap_ms=?, min_time_ms=?, merge_window_ms=? WHERE id=?');
            $st->execute([$name, $date, $gap, $minTime, $merge, int_field($in, 'id', 1, PHP_INT_MAX)]);
            $id = (int)$in['id'];
        } else {
            $st = $pdo->prepare('INSERT INTO events(name, date, pass_gap_ms, min_time_ms, merge_window_ms) VALUES(?,?,?,?,?)');
            $st->execute([$name, $date, $gap, $minTime, $merge]);
            $id = (int)$pdo->lastInsertId();
        }
        json_out(['ok' => true, 'id' => $id]);
    }

    if ($action === 'event_gun') {
        // {id, now:true} records the server time as the gun time; {id, gun_ms} sets it by hand; {id, gun_ms:null} clears it.
        $id = int_field($in, 'id', 1, PHP_INT_MAX);
        if (($in['now'] ?? false) === true) {
            $gun = now_ms();
        } elseif (array_key_exists('gun_ms', $in) && $in['gun_ms'] === null) {
            $gun = null;
        } else {
            $gun = int_field($in, 'gun_ms', 946684800000, 4102444800000);   // years 2000..2100
        }
        $pdo->prepare('UPDATE events SET gun_ms = ? WHERE id = ?')->execute([$gun, $id]);
        json_out(['ok' => true, 'gun_ms' => $gun]);
    }

    if ($action === 'event_end') {
        // {id, end:true} closes the event now; {id, end:false} reopens it. Passes after end_ms are not counted.
        $id = int_field($in, 'id', 1, PHP_INT_MAX);
        $end = ($in['end'] ?? false) === true ? now_ms() : null;
        $pdo->prepare('UPDATE events SET end_ms = ? WHERE id = ?')->execute([$end, $id]);
        json_out(['ok' => true, 'end_ms' => $end]);
    }

    if ($action === 'tp_save') {
        $eventId = int_field($in, 'event_id', 1, PHP_INT_MAX);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            json_out(['ok' => false, 'error' => 'timing point name is required'], 400);
        }
        $readerIds = $in['reader_ids'] ?? null;
        if (!is_array($readerIds) || !$readerIds) {
            json_out(['ok' => false, 'error' => 'choose at least one reader'], 400);
        }
        foreach ($readerIds as $r) {
            if (!is_int($r)) {
                json_out(['ok' => false, 'error' => 'reader_ids must be whole numbers'], 400);
            }
        }
        $readerIds = array_values(array_unique($readerIds));
        $tpId = isset($in['id']) ? int_field($in, 'id', 1, PHP_INT_MAX) : null;

        $pdo->beginTransaction();
        try {
            $known = $pdo->query('SELECT id FROM readers')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($readerIds as $r) {
                if (!in_array($r, array_map('intval', $known), true)) {
                    throw new InvalidArgumentException("unknown reader $r");
                }
            }
            // A reader may belong to only one timing point per event, otherwise it would be counted twice.
            $st = $pdo->prepare('SELECT tp.name, l.reader_id FROM timing_point_readers l '
                              . 'JOIN timing_points tp ON tp.id = l.timing_point_id '
                              . 'WHERE tp.event_id = ? AND tp.id IS NOT ?');
            $st->execute([$eventId, $tpId]);
            foreach ($st as $row) {
                if (in_array((int)$row['reader_id'], $readerIds, true)) {
                    throw new InvalidArgumentException("reader {$row['reader_id']} is already used by timing point \"{$row['name']}\" in this event");
                }
            }
            if ($tpId === null) {
                // Only finish timing for now; start/split kinds are in the schema for later.
                $seq = 1 + (int)$pdo->query('SELECT COALESCE(MAX(seq), 0) FROM timing_points WHERE event_id = ' . $eventId)->fetchColumn();
                $pdo->prepare("INSERT INTO timing_points(event_id, name, kind, seq) VALUES(?, ?, 'finish', ?)")
                    ->execute([$eventId, $name, $seq]);
                $tpId = (int)$pdo->lastInsertId();
            } else {
                $pdo->prepare('UPDATE timing_points SET name = ? WHERE id = ? AND event_id = ?')->execute([$name, $tpId, $eventId]);
                $pdo->prepare('DELETE FROM timing_point_readers WHERE timing_point_id = ?')->execute([$tpId]);
            }
            $ins = $pdo->prepare('INSERT INTO timing_point_readers(timing_point_id, reader_id) VALUES(?, ?)');
            foreach ($readerIds as $r) {
                $ins->execute([$tpId, $r]);
            }
            $pdo->commit();
        } catch (InvalidArgumentException $e) {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        json_out(['ok' => true, 'id' => $tpId]);
    }

    if ($action === 'tp_delete') {
        $id = int_field($in, 'id', 1, PHP_INT_MAX);
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM timing_point_readers WHERE timing_point_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM timing_points WHERE id = ?')->execute([$id]);
        $pdo->commit();
        json_out(['ok' => true]);
    }
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 503);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'database error: ' . $e->getMessage()], 500);
}
